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

/*
 * Feature: notifications wait in a queue and a worker delivers them.
 *
 * With the notification queue on, a poll only writes rows. A worker claims
 * the rows it will deliver, mails them, and records the outcome: a failure
 * is retried with a growing delay and a fifth failure is final. These
 * scenarios follow a notification from the row a poll writes to the update
 * the worker makes, and check the small rules each step relies on: who owns
 * a row, when a worker is considered dead, how long a retry waits.
 */

uses(TestCase::class);

// At file scope so the ST_* and STAT_* constants exist when the datasets are built.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * The rows thold wrote to the notification queue, by column.
 *
 * @return array<int, array<string, mixed>>
 */
function bdd_queue_inserts() {
	$rows = [];

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (strpos($call['sql'], 'INSERT INTO notification_queue') !== false) {
			$rows[] = array_combine(
				['topic', 'notification_list_id', 'object_id', 'object_name', 'host_id', 'hostname', 'event_time', 'event_data'],
				$call['params']
			);
		}
	}

	return $rows;
}

/**
 * A queued mail row as the worker reads it.
 *
 * @param int                  $id
 * @param int                  $attempts
 * @param array<string, mixed> $data
 *
 * @return array<string, mixed>
 */
function bdd_queue_mail_row($id, $attempts = 0, array $data = []) {
	return [
		'id'            => $id,
		'topic'         => 'thold_mail',
		'attempt_count' => $attempts,
		'event_data'    => json_encode($data + [
			'from'        => ['cacti@example.org', 'Cacti'],
			'to'          => 'ops@example.org',
			'cc'          => '',
			'bcc'         => 'audit@example.org',
			'replyto'     => '',
			'subject'     => 'ALERT: CPU',
			'body'        => '<body>Alert</body>',
			'body_text'   => 'Alert',
			'attachments' => [],
			'headers'     => [],
			'html'        => true,
		]),
	];
}

/**
 * Hand the threshold-notification drain these rows.
 *
 * @param array<int, array<string, mixed>> $rows
 *
 * @return void
 */
function bdd_queue_serve(array $rows) {
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', "topic NOT IN ('thold_dhost_mail'", $rows);
}

/**
 * The queue completion updates the worker issued, one entry per update.
 *
 * @return array<int, array{sql: string, params: array<int|string, mixed>}>
 */
function bdd_queue_completions() {
	return array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), static function ($call) {
		return strpos($call['sql'], 'UPDATE notification_queue') !== false
			&& (strpos($call['sql'], 'attempt_count = CASE') !== false || strpos($call['sql'], 'event_processed = 1') !== false);
	}));
}

/**
 * Queue one mail and return it.
 *
 * @param array<string, mixed> $args
 *
 * @return array<string, mixed>
 */
function bdd_queue_mail(array $args = []) {
	CactiStubs::$configOptions['thold_notification_queue'] = 'on';
	CactiStubs::$configOptions += ['thold_from_email' => 'cacti@example.org', 'thold_from_name' => 'Cacti Alerts'];

	$args += [
		'to'      => 'ops@example.org',
		'bcc'     => 'audit@example.org',
		'from'    => '',
		'subject' => 'ALERT: CPU',
		'message' => 'Body',
		'files'   => [],
		'host'    => ['id' => 2, 'hostname' => '10.0.0.1'],
	];

	thold_mail($args['to'], $args['bcc'], $args['from'], $args['subject'], $args['message'], $args['files'], [], 9, $args['host']);

	return bdd_queue_inserts();
}

describe('Feature: a failed delivery is retried later with a growing delay', function () {
	test('the wait doubles with every failed attempt up to an hour', function ($attempt, $seconds) {
		// Given a delivery that has failed this many times
		// When the retry delay is computed
		// Then it is a minute doubled once per earlier failure, never more than an hour
		expect(thold_notification_retry_delay($attempt))->toBe($seconds);
	})->with([
		'the third failure waits four minutes'    => [3, 240],
		'the fifth failure waits sixteen minutes' => [5, 960],
		'the eighth failure is capped at an hour' => [8, 3600],
		'a huge attempt count is still an hour'   => [64, 3600],
		'a count held as text'                    => ['4', 480],
	]);

	test('a failed delivery is rescheduled and released for the next claim until the fifth failure', function ($previous, $retried, $attempt, $delay) {
		// Given a row that has failed this many times before
		// When another failure is recorded
		thold_notification_record_delivery(42, 77, 'smtp down', 0.5, $previous);
		$update = bdd_queue_completions()[0]['params'];

		// Then the attempt is counted and, before the fifth, the row is released with a delay
		expect($update[3])->toBe($attempt);

		if ($retried) {
			expect($update[5])->toBe($delay)
				->and($update[8])->toBe(0);
		} else {
			expect($update[7])->toBe(1);
		}
	})->with([
		'after one earlier failure'           => [1, true, 2, 120],
		'after three earlier failures'        => [3, true, 4, 480],
		'after four earlier failures it ends' => [4, false, 5, null],
		'after many earlier failures it ends' => [10, false, 11, null],
		'with a negative count it starts over' => [-3, true, 1, 60],
		'with no count it starts over'        => [null, true, 1, 60],
	]);

	test('a delivery that finally succeeds is counted and finished', function ($previous, $attempt) {
		// Given a row that failed before
		// When it is delivered
		thold_notification_record_delivery(42, 77, '', 0.5, $previous);
		$update = bdd_queue_completions()[0]['params'];

		// Then the success is attempt number previous + 1, flagged done with no error
		expect($update[0])->toBe(0)
			->and($update[1])->toBe('')
			->and($update[3])->toBe($attempt)
			->and($update[7])->toBe(1);
	})->with([
		'after four failures'  => [4, 5],
		'after one failure'    => [1, 2],
		'on the first attempt' => [0, 1],
	]);

	test('nothing is recorded for a worker without an id or a batch without valid rows', function ($records, $pid) {
		// Given a batch the worker cannot own
		// When it is recorded
		$result = thold_notification_record_deliveries($records, $pid, 'smtp down', 0.5);

		// Then there is nothing to update and no failure is reported
		expect($result)->toBeTrue()
			->and(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	})->with([
		'a worker id of zero'     => [[42 => 0], 0],
		'a negative worker id'    => [[42 => 0], -5],
		'only a row id of zero'   => [[0 => 0], 77],
		'only a negative row id'  => [[-7 => 1], 77],
	]);

	test('a bad row id in a batch is skipped without hiding the good ones', function () {
		// Given a batch with one bad row id and one good one
		CactiStubs::willReturn('db_affected_rows', 1);

		// When the batch is recorded
		thold_notification_record_deliveries([-1 => 0, 55 => 2], 77, 'smtp down', 0.5);
		$update = bdd_queue_completions()[0]['params'];

		// Then only the good row is updated, with its next attempt number
		expect(array_slice($update, -2))->toBe([55, 77])
			->and($update[2])->toBe(55)
			->and($update[3])->toBe(3);
	});

	test('a mixed batch retries the young failures and ends the old ones together', function () {
		// Given one row on its first failure and one on its fifth
		CactiStubs::willReturn('db_affected_rows', 2);

		// When both fail again
		thold_notification_record_deliveries([61 => 0, 62 => 4], 77, 'smtp down', 0.5);
		$update = bdd_queue_completions()[0]['params'];

		// Then the first is rescheduled and the second is final in the same statement
		expect(array_slice($update, 2, 4))->toBe([61, 1, 62, 5])
			->and(array_slice($update, 6, 3))->toBe([61, 60, 62])
			->and(bdd_queue_completions()[0]['sql'])->toContain('THEN FROM_UNIXTIME')
			->and(bdd_queue_completions()[0]['sql'])->toContain('THEN NULL');
	});

	test('the error text recorded with a failure is one bounded line', function ($error, $recorded) {
		// Given a delivery error
		// When it is recorded
		thold_notification_record_delivery(42, 77, $error, 0.5);

		// Then the stored text has no line breaks and fits the column
		expect(bdd_queue_completions()[0]['params'][1])->toBe($recorded);
	})->with([
		'unix line breaks'    => ["first\nsecond", 'first second'],
		'windows line breaks' => ["first\r\nsecond", 'first  second'],
		'a long message'      => [str_repeat('a', 129), str_repeat('a', 128)],
		'an exact fit'        => [str_repeat('b', 128), str_repeat('b', 128)],
		'multibyte text'      => [str_repeat('é', 130), str_repeat('é', 128)],
	]);
});

describe('Feature: the queue page shows where each notification stands', function () {
	test('the status cells describe a row by its progress', function (array $row, array $expected) {
		// Given a queue row
		// When its cells are built
		$cells = thold_notification_queue_status_cells($row);

		// Then each cell says what the operator needs to know
		expect($cells)->toBe($expected);
	})->with([
		'a delivered row' => [
			['event_processed' => 1, 'error_code' => 0, 'attempt_count' => 1, 'next_attempt' => null, 'event_processed_runtime' => 1.5],
			['event_processed' => 'Done', 'error_code' => 'Success', 'attempt_count' => 1, 'next_attempt' => 'N/A', 'event_processed_runtime' => '1.50'],
		],
		'a failed final row' => [
			['event_processed' => 1, 'error_code' => 3, 'attempt_count' => 5, 'next_attempt' => '', 'event_processed_runtime' => 0],
			['event_processed' => 'Done', 'error_code' => 'Errored', 'attempt_count' => 5, 'next_attempt' => 'N/A', 'event_processed_runtime' => '0.00'],
		],
		'a row waiting for a retry' => [
			['event_processed' => 0, 'error_code' => 1, 'attempt_count' => 2, 'next_attempt' => '2026-01-01 10:04:00', 'event_processed_runtime' => 0.3],
			['event_processed' => 'Pending', 'error_code' => 'N/A', 'attempt_count' => 2, 'next_attempt' => '2026-01-01 10:04:00', 'event_processed_runtime' => 'N/A'],
		],
		'a row not yet tried' => [
			['event_processed' => 0],
			['event_processed' => 'Pending', 'error_code' => 'N/A', 'attempt_count' => 0, 'next_attempt' => 'N/A', 'event_processed_runtime' => 'N/A'],
		],
		'counts held as text' => [
			['event_processed' => '1', 'error_code' => '2', 'attempt_count' => '3'],
			['event_processed' => 'Done', 'error_code' => 'Errored', 'attempt_count' => 3, 'next_attempt' => 'N/A', 'event_processed_runtime' => '0.00'],
		],
		'a finished row with no error code' => [
			['event_processed' => 1],
			['event_processed' => 'Done', 'error_code' => 'Success', 'attempt_count' => 0, 'next_attempt' => 'N/A', 'event_processed_runtime' => '0.00'],
		],
	]);
});

describe('Feature: a worker knows whether a colleague is still alive', function () {
	test('a worker is stale once its last sign of life is older than the timeout', function (array $process, $timeout, $stale) {
		// Given a worker row and a timeout
		// When staleness is judged
		// Then only a heartbeat at least one timeout old counts
		expect(thold_notification_process_is_stale($process, $timeout))->toBe($stale);
	})->with([
		'exactly one timeout old'              => [['heartbeat_at' => 700, 'current_timestamp' => 1000], 300, true],
		'one second short of the timeout'      => [['heartbeat_at' => 701, 'current_timestamp' => 1000], 300, false],
		'only a start time to go on'           => [['started_at' => 100, 'current_timestamp' => 1000], 300, true],
		'a fresh heartbeat beats an old start' => [['started_at' => 100, 'heartbeat_at' => 900, 'current_timestamp' => 1000], 300, false],
		'a zero timeout counts as one second'  => [['heartbeat_at' => 999, 'current_timestamp' => 1000], 0, true],
		'a negative timeout counts as one second' => [['heartbeat_at' => 1000, 'current_timestamp' => 1000], -5, false],
		'no timestamps at all'                 => [['current_timestamp' => 1000], 300, false],
		'a heartbeat from the future'          => [['heartbeat_at' => 1200, 'current_timestamp' => 1000], 300, false],
		'a timeout held as text'               => [['heartbeat_at' => 700, 'current_timestamp' => 1000], '300', true],
	]);

	test('without a clock reading the present time is used', function () {
		// Given a worker that last beat long ago and no clock reading in the row
		$process = ['heartbeat_at' => time() - 10000];

		// When staleness is judged
		// Then the real clock makes it stale
		expect(thold_notification_process_is_stale($process, 300))->toBeTrue();
	});

	test('a live process is the registered worker unless it is younger than its row', function ($registered, $now, $age, $same) {
		// Given a process row created at $registered and a process of this age
		$elapsed = static function () use ($age) {
			return $age;
		};

		// When identity is checked
		// Then a process younger than its row (plus five seconds of slack) is a reused pid
		expect(thold_notification_process_matches(42, $registered, $now, $elapsed))->toBe($same);
	})->with([
		'a process exactly as old as its row'  => [500, 1000, 500, true],
		'a process older than its row'         => [500, 1000, 4000, true],
		'a process a little younger'           => [500, 1000, 496, true],
		'a process far younger'                => [500, 1000, 10, false],
		'age that is not a whole number'       => [500, 1000, '600', null],
		'a negative age'                       => [500, 1000, -1, null],
		'a row from the future'                => [500, 400, 600, null],
		'a row with no registration time'      => [0, 1000, 600, null],
	]);

	test('a pid that is not positive can never be matched', function ($pid) {
		// Given a pid that is zero or negative
		// When identity is checked
		// Then there is nothing to verify
		expect(thold_notification_process_matches($pid, 500, 1000, static function () {
			return 600;
		}))->toBeNull();
	})->with([
		'zero'     => [0],
		'negative' => [-4],
	]);

	test('the age of a process is the first answer ps can give', function () {
		// Given a runner that answers the seconds field at once
		$asked  = [];
		$runner = static function ($field, $pid) use (&$asked) {
			$asked[] = $field;

			return [0, ['  90']];
		};

		// When the age is read
		// Then the portable field is not needed
		expect(thold_notification_probe_elapsed(42, $runner))->toBe(90)
			->and($asked)->toBe(['etimes']);
	});

	test('a runner that prints nothing sends the probe to the portable field', function () {
		// Given a runner whose first answer has no output lines
		$runner = static function ($field, $pid) {
			return $field === 'etimes' ? [0, []] : [0, ['1-00:00:01']];
		};

		// When the age is read
		// Then the portable field supplies it
		expect(thold_notification_probe_elapsed(42, $runner))->toBe(86401);
	});

	test('the elapsed time of ps is read in every format it prints', function ($text, $seconds) {
		// Given the text ps prints
		// When it is parsed
		// Then it is seconds, or false when it cannot be read
		expect(thold_notification_elapsed_seconds($text))->toBe($seconds);
	})->with([
		'minutes and seconds only'        => ['00:05', 5],
		'hours minutes and seconds'       => ['1:00:00', 3600],
		'days hours minutes and seconds'  => ['2-00:00:00', 172800],
		'days with minutes and seconds'   => ['10-05:00', 864300],
		'whitespace around plain seconds' => [' 42 ', 42],
		'an empty answer'                 => ['', false],
		'too many fields'                 => ['1:2:3:4', false],
		'a negative number'               => ['-5', false],
	]);

	test('a worker lease is held only when the database says one', function ($method, $answer, $held) {
		// Given the database's answer to the lease query
		CactiStubs::willReturn('db_fetch_cell_prepared', $answer);

		// When the lease is asked for
		// Then only a one means the lease is held
		expect($method(2))->toBe($held);
	})->with([
		'acquired'                    => ['thold_notification_acquire_lock', '1', true],
		'held by another worker'      => ['thold_notification_acquire_lock', '0', false],
		'a failed acquire query'      => ['thold_notification_acquire_lock', false, false],
		'owned by this connection'    => ['thold_notification_owns_lock', '1', true],
		'owned by another connection' => ['thold_notification_owns_lock', '0', false],
		'not owned by anyone'         => ['thold_notification_owns_lock', null, false],
		'released'                    => ['thold_notification_release_lock', '1', true],
		'not held, so not released'   => ['thold_notification_release_lock', null, false],
	]);

	test('each worker slot has its own lease name', function ($thread, $name) {
		// Given a worker slot
		// When its lease is named
		// Then the name carries the slot as a number
		expect(thold_notification_lock_name($thread))->toBe($name);
	})->with([
		'a numeric slot'    => [7, 'thold_notify_child_7'],
		'a slot held as text' => ['3', 'thold_notify_child_3'],
		'a slot that is not a number' => ['abc', 'thold_notify_child_0'],
	]);
});

describe('Feature: a worker owns the rows it claims', function () {
	test('a worker id that is not positive claims nothing', function ($pid) {
		// Given an invalid worker id
		// When it claims rows
		$claimed = thold_notification_claim($pid);

		// Then no row is touched
		expect($claimed)->toBe(0)
			->and(CactiStubs::$calls)->toBe([]);
	})->with([
		'zero'     => [0],
		'negative' => [-3],
		'text'     => ['abc'],
	]);

	test('the claim stamps the worker id as a number on unowned rows only', function () {
		// Given a worker id held as text
		CactiStubs::willReturn('db_affected_rows', 4);

		// When it claims rows
		$claimed = thold_notification_claim('12');

		// Then the update carries the number and reports how many rows were taken
		$updates = CactiStubs::callsTo('db_execute_prepared');

		expect($claimed)->toBe(4)
			->and($updates[0]['params'])->toBe([12])
			->and($updates[0]['sql'])->toContain('AND process_id = 0');
	});

	test('rows owned by a worker that no longer exists are freed before the claim', function () {
		// Given an unprocessed row owned by a process that is gone
		CactiStubs::willReturn('db_fetch_cell_prepared', 1);

		// When a worker claims
		thold_notification_claim(77);

		// Then the orphan is released first, then the unowned rows are claimed
		$updates = CactiStubs::callsTo('db_execute_prepared');

		expect($updates)->toHaveCount(2)
			->and($updates[0]['sql'])->toContain('SET nq.process_id = 0')
			->and($updates[1]['params'])->toBe([77]);
	});

	test('releasing a claim reports whether the database accepted it', function ($accepted) {
		// Given the database accepts or refuses the release
		CactiStubs::willReturn('db_execute_prepared', $accepted);

		// When a worker releases its rows
		// Then the answer is passed on
		expect(thold_notification_release_claim(77))->toBe($accepted);
	})->with([
		'accepted' => [true],
		'refused'  => [false],
	]);

	test('a worker id that is not positive has nothing to release', function ($pid) {
		// Given an invalid worker id
		// When it releases its rows
		// Then that succeeds without touching the queue
		expect(thold_notification_release_claim($pid))->toBeTrue()
			->and(CactiStubs::$calls)->toBe([]);
	})->with([
		'zero'     => [0],
		'negative' => [-1],
	]);

	test('a terminal update succeeds only while the worker still owns every row', function ($ids, $affected) {
		// Given an update that touched this many rows
		CactiStubs::willReturn('db_affected_rows', $affected);

		// When it is completed for these row ids
		$done = thold_notification_complete('UPDATE notification_queue SET event_processed = 1 WHERE id IN (?)', [1], $ids, 77);

		// Then it is accepted when at least as many rows changed as were expected
		expect($done)->toBeTrue();
	})->with([
		'one row, one changed'            => [[91], 1],
		'two rows, two changed'           => [[91, 92], 2],
		'more changed than expected'      => [[91], 3],
		'ids held as text'                => [['91', '92'], 2],
		'a zero id is not a row'          => [[91, 0], 1],
		'text that is not an id is dropped' => [[91, 'x'], 1],
	]);

	test('a completion that lost its rows aborts and says which worker lost which rows', function () {
		// Given an update that touched fewer rows than expected
		CactiStubs::willReturn('db_affected_rows', 1);

		// When it is completed
		$error = null;

		try {
			thold_notification_complete('UPDATE notification_queue SET event_processed = 1', [1], [91, 92, 93], 78);
		} catch (RuntimeException $e) {
			$error = $e->getMessage();
		}

		// Then the failure names both
		expect($error)->toContain('process 78')->and($error)->toContain('91, 92, 93');
	});
});

describe('Feature: a queued notification keeps what the worker needs to deliver it', function () {
	test('the row names its topic, list, object and device', function () {
		// Given a mail for threshold 12 on a device
		$data = ['subject' => 'ALERT: CPU', 'data' => ['id' => 12, 'name' => 'CPU load'], 'to' => 'ops@example.org'];
		$host = ['id' => 4, 'hostname' => '10.0.0.4', 'description' => 'edge-1'];

		// When it is queued on list 3
		thold_notification_add('thold_mail', $data, 'id', 3, $host);
		$row = bdd_queue_inserts()[0];

		// Then the row carries each fact in its own column
		expect($row)->toMatchArray([
			'topic'                => 'thold_mail',
			'notification_list_id' => 3,
			'object_id'            => 12,
			'object_name'          => 'CPU load',
			'host_id'              => 4,
			'hostname'             => '10.0.0.4',
		]);
	});

	test('the payload is stored as JSON that decodes to what was queued', function () {
		// Given a payload with accents and nesting
		$data = ['subject' => 'Température élevée', 'data' => ['id' => 1], 'headers' => ['X-Mailer' => 'thold']];
		$host = [];

		// When it is queued
		thold_notification_add('thold_mail', $data, 'id', 0, $host);

		// Then the stored text decodes back to the same payload
		expect(json_decode(bdd_queue_inserts()[0]['event_data'], true))->toBe($data);
	});

	test('the object is named after the first of its name, description or subject', function ($data, $name) {
		// Given a payload with some of the naming fields
		$host = [];

		// When it is queued
		thold_notification_add('thold_mail', $data, 'id', 0, $host);

		// Then the row is named after the most specific one
		expect(bdd_queue_inserts()[0]['object_name'])->toBe($name);
	})->with([
		'a name'                  => [['subject' => 'S', 'data' => ['id' => 1, 'name' => 'N', 'description' => 'D']], 'N'],
		'a description'           => [['subject' => 'S', 'data' => ['id' => 1, 'description' => 'D']], 'D'],
		'only a subject'          => [['subject' => 'S', 'data' => ['id' => 1]], 'S'],
	]);

	test('an unnamed object is stored with the placeholder name spelled correctly', function () {
		// Given a payload with no name, description or subject
		$data = ['data' => ['id' => 1]];
		$host = [];

		// When it is queued
		thold_notification_add('thold_cmd', $data, 'id', 0, $host);

		// Then the placeholder reads "Not Specified"
		expect(bdd_queue_inserts()[0]['object_name'])->toBe('Not Specified');
	});

	test('the object id is read from the key the caller names', function ($key, $id) {
		// Given a payload with two possible id fields
		$data = ['data' => ['id' => 5, 'thold_id' => 9]];
		$host = [];

		// When it is queued with this key
		thold_notification_add('thold_mail', $data, $key, 0, $host);

		// Then the object id is the one under that key, or zero when it is absent
		expect(bdd_queue_inserts()[0]['object_id'])->toBe($id);
	})->with([
		'the default key'    => ['id', 5],
		'another key'        => ['thold_id', 9],
		'a key that is absent' => ['missing', 0],
	]);

	test('a device that is localhost is shown by its description', function ($host, $hostname, $hostId) {
		// Given a device
		$data = ['data' => ['id' => 1]];

		// When a notification for it is queued
		thold_notification_add('thold_mail', $data, 'id', 0, $host);

		// Then the row names the device sensibly
		$row = bdd_queue_inserts()[0];

		expect($row['hostname'])->toBe($hostname)
			->and($row['host_id'])->toBe($hostId);
	})->with([
		'localhost'            => [['id' => 1, 'hostname' => 'localhost', 'description' => 'Cacti Server'], 'Cacti Server', 1],
		'an address'           => [['id' => 8, 'hostname' => '10.1.1.1', 'description' => 'edge'], '10.1.1.1', 8],
		'no device at all'     => [[], 'unknown', 0],
	]);

	test('a list id held as text is stored as a number', function () {
		// Given a list id from a text column
		$data = ['data' => ['id' => 1]];
		$host = [];

		// When it is queued
		thold_notification_add('thold_mail', $data, 'id', '3', $host);

		// Then the column holds the number
		expect(bdd_queue_inserts()[0]['notification_list_id'])->toBe(3);
	});

	test('the row is stamped with the time it was queued', function () {
		// Given any notification
		$data = ['data' => ['id' => 1]];
		$host = [];

		// When it is queued
		$before = time();
		thold_notification_add('thold_mail', $data, 'id', 0, $host);
		$after = time();

		// Then the event time is a database timestamp from this moment
		$stamp = strtotime(bdd_queue_inserts()[0]['event_time']);

		expect(bdd_queue_inserts()[0]['event_time'])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/')
			->and($stamp)->toBeGreaterThanOrEqual($before)
			->and($stamp)->toBeLessThanOrEqual($after);
	});
});

describe('Feature: a mail is queued with its sender, recipients and attachments', function () {
	test('the sender is the configured address and name unless the caller gives one', function ($from, array $options, array $expected) {
		// Given sender settings and a caller sender
		CactiStubs::$configOptions = $options + CactiStubs::$configOptions;

		// When a mail is queued
		$mail = json_decode(bdd_queue_mail(['from' => $from])[0]['event_data'], true);

		// Then the sender is the one the rules pick
		expect($mail['from'])->toBe($expected);
	})->with([
		'the configured address and name'      => ['', [], ['cacti@example.org', 'Cacti Alerts']],
		'a configured address without a name'  => ['', ['thold_from_name' => ''], ['cacti@example.org', 'Cacti']],
		'a caller sender has no display name'  => ['noc@example.org', [], ['noc@example.org', '']],
	]);

	test('with no sender configured the mail comes from cacti at the host name', function () {
		// Given no configured sender and a known host name
		$previous            = $_SERVER['HOSTNAME'] ?? null;
		$_SERVER['HOSTNAME'] = 'monitor1';
		CactiStubs::$configOptions['thold_from_email'] = '';

		try {
			// When a mail is queued
			$mail = json_decode(bdd_queue_mail()[0]['event_data'], true);
		} finally {
			if ($previous === null) {
				unset($_SERVER['HOSTNAME']);
			} else {
				$_SERVER['HOSTNAME'] = $previous;
			}
		}

		// Then the sender is built from the host name
		expect($mail['from'][0])->toBe('cacti@monitor1');
	});

	test('the recipients, subject and list are queued as given', function () {
		// Given a mail with a bcc
		// When it is queued on list 9
		$row = bdd_queue_mail(['subject' => ' ALERT: CPU ']);

		// Then the topic, list and addresses are in the row
		$mail = json_decode($row[0]['event_data'], true);

		expect($row)->toHaveCount(1)
			->and($row[0]['topic'])->toBe('thold_mail')
			->and($row[0]['notification_list_id'])->toBe(9)
			->and($mail['to'])->toBe('ops@example.org')
			->and($mail['bcc'])->toBe('audit@example.org')
			->and($mail['subject'])->toBe('ALERT: CPU');
	});

	test('a queued mail is named after its subject', function () {
		// Given a mail, which carries no object name of its own
		// When it is queued
		$row = bdd_queue_mail(['subject' => 'ALERT: CPU']);

		// Then the queue page lists it by its subject
		expect($row[0]['object_name'])->toBe('ALERT: CPU');
	});

	test('the object of a queued mail is the threshold when it is named, else the device', function ($host, $id) {
		// Given a device row, with or without a threshold id
		// When a mail is queued
		$row = bdd_queue_mail(['host' => $host]);

		// Then the Object ID column holds the id the mail was built with
		expect($row[0]['object_id'])->toBe($id);
	})->with([
		'a threshold id on the row' => [['id' => 2, 'thold_id' => 41], 41],
		'only a device id'          => [['id' => 2], 2],
	]);

	test('a different topic is queued when the caller asks for one', function () {
		// Given a device mail
		CactiStubs::$configOptions['thold_notification_queue'] = 'on';
		$host = ['id' => 2];

		// When it is queued under the device-down topic
		thold_mail('ops@example.org', '', '', 'Down', 'Body', [], [], 0, $host, '', 7, 'thold_dhost_mail');

		// Then the row carries that topic
		expect(bdd_queue_inserts()[0]['topic'])->toBe('thold_dhost_mail');
	});

	test('a graph is attached as an encoded image only when the body asks for it', function ($message, $attached) {
		// Given a mail with a graph descriptor
		$files = ['local_graph_id' => 7, 'local_data_id' => 4];

		// When it is queued
		$mail = json_decode(bdd_queue_mail(['message' => $message, 'files' => $files])[0]['event_data'], true);

		// Then the graph travels with it only when the body has a graph token
		if ($attached) {
			expect($mail['attachments'])->toHaveCount(1)
				->and($mail['attachments'][0]['filename'])->toBe('graph_7.png')
				->and($mail['attachments'][0]['mime_type'])->toBe('image/png')
				->and($mail['attachments'][0]['local_data_id'])->toBe(4)
				->and(base64_decode($mail['attachments'][0]['attachment'], true))->toStartWith("\x89PNG");
		} else {
			expect($mail['attachments'])->toBeNull();
		}
	})->with([
		'a body with a graph token'    => ['See <GRAPH>', true],
		'a body without a graph token' => ['No picture', false],
	]);

	test('every graph in a list is attached', function () {
		// Given two graphs and a body that wants them
		$files = [
			['local_graph_id' => 7, 'local_data_id' => 4],
			['local_graph_id' => 8, 'local_data_id' => 5],
		];

		// When the mail is queued
		$mail = json_decode(bdd_queue_mail(['message' => '<GRAPH>', 'files' => $files])[0]['event_data'], true);

		// Then both are attached in order
		expect(array_column($mail['attachments'], 'filename'))->toBe(['graph_7.png', 'graph_8.png']);
	});

	test('sending separately queues one row per valid address and logs the invalid ones', function () {
		// Given a list with a padded address, an invalid one and a trailing comma
		CactiStubs::$configOptions['thold_send_email_separately'] = 'on';

		// When the mail is queued
		$rows = bdd_queue_mail(['to' => 'a@example.org, b@example.org, not-an-address,']);

		// Then each valid address has its own row and the bad one is reported
		expect(array_map(static function ($row) {
			return json_decode($row['event_data'], true)['to'];
		}, $rows))->toBe(['a@example.org', 'b@example.org'])
			->and(CactiStubs::$log)->toContain("WARNING: Not sending Email to invalid address 'not-an-address' Subject:ALERT: CPU");
	});

	test('mail sent separately straight away still reaches the bcc recipients', function () {
		// Given separate mail with a bcc, sent without the queue
		CactiStubs::$configOptions['thold_send_email_separately'] = 'on';
		CactiStubs::$configOptions['thold_from_email']            = 'cacti@example.org';
		$host                                                     = ['id' => 2];

		// When it is sent
		thold_mail('a@example.org,b@example.org', 'audit@example.org', '', 'ALERT: CPU', 'Body', [], [], 0, $host);

		// Then the bcc address is on at least one of the mails, as it is when the same mail is queued
		expect(array_filter(array_column(CactiStubs::$mail, 'bcc')))->not->toBe([]);
	});

	test('a mail sent straight away is not queued', function () {
		// Given the queue is off
		CactiStubs::$configOptions['thold_from_email'] = 'cacti@example.org';
		$host                                          = ['id' => 2];

		// When a mail is sent
		thold_mail('ops@example.org', 'audit@example.org', '', 'ALERT: CPU', 'Body', [], [], 0, $host);

		// Then the mailer got it and the queue did not
		expect(CactiStubs::$mail)->toHaveCount(1)
			->and(CactiStubs::$mail[0]['bcc'])->toBe('audit@example.org')
			->and(bdd_queue_inserts())->toBe([]);
	});
});

describe('Feature: a worker delivers the queued mail', function () {
	test('a queued mail is sent to its recipients and recorded as delivered', function () {
		// Given a claimed mail on its first attempt
		bdd_queue_serve([bdd_queue_mail_row(31)]);

		// When the worker drains the queue
		process_non_device_notifications(77, 'all', 0);

		// Then it was mailed and the row is finished with attempt one and no error
		$update = bdd_queue_completions()[0]['params'];

		expect(CactiStubs::$mail)->toHaveCount(1)
			->and(CactiStubs::$mail[0]['to'])->toBe('ops@example.org')
			->and(CactiStubs::$mail[0]['bcc'])->toBe('audit@example.org')
			->and(CactiStubs::$mail[0]['subject'])->toBe('ALERT: CPU')
			->and($update[0])->toBe(0)
			->and($update[3])->toBe(1);
	});

	test('every claimed mail is delivered in the order it was queued', function () {
		// Given two claimed mails
		bdd_queue_serve([
			bdd_queue_mail_row(31, 0, ['subject' => 'first']),
			bdd_queue_mail_row(32, 0, ['subject' => 'second']),
		]);

		// When the worker drains the queue
		process_non_device_notifications(77, 'all', 0);

		// Then both were mailed in order and each has its own completion
		expect(array_column(CactiStubs::$mail, 'subject'))->toBe(['first', 'second'])
			->and(bdd_queue_completions())->toHaveCount(2);
	});

	test('a mail the mailer refuses is logged and scheduled for another try', function () {
		// Given a mailer that reports an error
		bdd_queue_serve([bdd_queue_mail_row(31, 1)]);
		CactiStubs::willReturn('mailer', 'connection refused');

		// When the worker drains the queue
		process_non_device_notifications(77, 'all', 0);

		// Then the failure is logged and the row waits two minutes
		$update = bdd_queue_completions()[0]['params'];

		expect(CactiStubs::$log)->toContain("ERROR: Sending Email Failed To:ops@example.org Subject:ALERT: CPU.  Error was:'connection refused'")
			->and($update[0])->toBe(1)
			->and($update[1])->toBe('connection refused')
			->and($update[5])->toBe(120);
	});

	test('a mail on its fifth failure is not retried again', function () {
		// Given a mail that already failed four times and fails again
		bdd_queue_serve([bdd_queue_mail_row(31, 4)]);
		CactiStubs::willReturn('mailer', 'connection refused');

		// When the worker drains the queue
		process_non_device_notifications(77, 'all', 0);

		// Then the row is finished with its error
		$update = bdd_queue_completions()[0]['params'];

		expect($update[3])->toBe(5)
			->and($update[7])->toBe(1)
			->and(bdd_queue_completions()[0]['sql'])->not->toContain('FROM_UNIXTIME');
	});

	test('an operator who suspended notifications stops the drain before any mail', function () {
		// Given an operator suspension and a claimed mail
		CactiStubs::$configOptions['thold_notification_suspended'] = 1;
		bdd_queue_serve([bdd_queue_mail_row(31)]);

		// When the worker drains the queue
		process_non_device_notifications(77, 'all', 0);

		// Then nothing is mailed or recorded and the operator is reminded once
		expect(CactiStubs::$mail)->toBe([])
			->and(bdd_queue_completions())->toBe([])
			->and(CactiStubs::callsTo('debounce_run_notification'))->toHaveCount(1);
	});

	test('a worker that started suspended does not read the queue rows at all', function () {
		// Given notifications were already suspended when the worker started
		bdd_queue_serve([bdd_queue_mail_row(31)]);

		// When the worker drains the queue
		process_non_device_notifications(77, 'all', 1);

		// Then nothing is mailed and the reminder is raised
		expect(CactiStubs::$mail)->toBe([])
			->and(CactiStubs::callsTo('debounce_run_notification'))->toHaveCount(1);
	});

	test('a missing field in a queued mail is delivered as empty rather than aborting the drain', function () {
		// Given a queued mail whose payload lacks its reply-to and headers
		$row               = bdd_queue_mail_row(31);
		$data              = json_decode($row['event_data'], true);
		unset($data['replyto'], $data['headers'], $data['cc']);
		$row['event_data'] = json_encode($data);
		bdd_queue_serve([$row]);

		// When the worker drains the queue
		process_non_device_notifications(77, 'all', 0);

		// Then the mail still goes out
		expect(CactiStubs::$mail)->toHaveCount(1);
	});
});

describe('Feature: a poll queues an alert and a worker mails it', function () {
	test('the alert a poll queued is the alert the worker mails', function () {
		// Given the queue is on and a threshold with an alert recipient
		CactiStubs::$configOptions['thold_notification_queue'] = 'on';
		CactiStubs::$configOptions['thold_from_email']         = 'cacti@example.org';

		// When the threshold alerts
		ThresholdScenario::threshold(['thold_hi' => 90, 'lastread' => 95])->alertRecipient('ops@example.org')->poll();

		// Then nothing is sent by the poll itself and one row is waiting
		$rows = bdd_queue_inserts();

		expect(CactiStubs::$mail)->toBe([])
			->and($rows)->toHaveCount(1)
			->and($rows[0]['topic'])->toBe('thold_mail');

		// When a worker later drains the row
		CactiStubs::reset();
		bdd_queue_serve([['id' => 31, 'topic' => 'thold_mail', 'attempt_count' => 0, 'event_data' => $rows[0]['event_data']]]);
		process_non_device_notifications(77, 'all', 0);

		// Then the recipient gets the subject the poll composed
		expect(CactiStubs::$mail)->toHaveCount(1)
			->and(CactiStubs::$mail[0]['to'])->toStartWith('ops@example.org')
			->and(CactiStubs::$mail[0]['subject'])->toBe('ALERT: CPU utilisation went above Threshold of 90.00 with 95.00');
	});
});

describe('Feature: malformed command notifications do not stop delivery', function () {
	test('a bad threshold command fails once and the next mail is delivered', function ($event) {
		bdd_queue_serve([
			['id' => 31, 'topic' => 'thold_cmd', 'event_data' => $event],
			bdd_queue_mail_row(32),
		]);

		process_non_device_notifications(77, 'all', 0);

		$updates = bdd_queue_completions();
		expect($updates)->toHaveCount(2)
			->and($updates[0]['sql'])->toContain('event_processed = 1')->toContain('AND process_id = ?')
			->and($updates[0]['params'][0])->toBe(1)
			->and($updates[0]['params'][1])->toBe('Invalid command notification data')
			->and(array_slice($updates[0]['params'], -2))->toBe([31, 77])
			->and(array_slice($updates[1]['params'], -2))->toBe([32, 77])
			->and(CactiStubs::$mail)->toHaveCount(1);
	})->with([
		'empty payload'              => [''],
		'invalid JSON'               => ['{'],
		'blank command'              => ['{"command":"  ","data":{"id":1},"environment":[]}'],
		'command with a null byte'   => ['{"command":"true\u0000","data":{"id":1},"environment":[]}'],
		'missing row'                => ['{"command":"true","environment":[]}'],
		'missing ID'                 => ['{"command":"true","data":{},"environment":[]}'],
		'malformed environment'      => ['{"command":"true","data":{"id":1},"environment":[[]]}'],
	]);

	test('an invalid device command is completed only by the worker that claimed it', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [
			['id' => 41, 'topic' => 'thold_dhost_cmd', 'event_data' => 'null'],
			['id' => 42, 'topic' => 'thold_uhost_cmd', 'event_data' => '{"command":"true","data":{"id":"7"}}'],
		]);

		process_device_notifications(88, 'all', 0);

		$updates = bdd_queue_completions();
		expect($updates)->toHaveCount(2)
			->and($updates[0]['params'][0])->toBe(1)
			->and(array_slice($updates[0]['params'], -2))->toBe([41, 88])
			->and($updates[1]['params'][0])->toBe(0)
			->and(array_slice($updates[1]['params'], -2))->toBe([42, 88]);
	});

	test('logging command output tolerates a missing source row', function ($data) {
		$output = [];

		thold_process_command_output($output, 1, 'thold_cmd', $data);

		expect(CactiStubs::$log[0])->toContain('Missing object ID');
	})->with([[''], [[]]]);
});
